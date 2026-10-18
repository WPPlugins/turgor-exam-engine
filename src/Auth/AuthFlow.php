<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One entry point for a submitted auth form, shared by the page
 * (AuthPage) and the popup (AuthRest). Resetting a password is not here: its
 * link always lands on the page, which handles it itself.
 */
final class AuthFlow
{
    public const VIEWS = ['login', 'signup', 'forgot'];

    /**
     * @param array<string, mixed> $data
     */
    public static function submit(string $view, array $data): AuthResult
    {
        // An add-on's gate (a captcha, say) runs before anything is looked up
        // or attempted. A WP_Error refuses the submit with its own message.
        $blocked = apply_filters('turgee_auth_precheck', null, $view, $data);

        if ($blocked instanceof \WP_Error) {
            return AuthResult::fail(wp_strip_all_tags($blocked->get_error_message()));
        }

        return match ($view) {
            'login'  => Login::attempt($data),
            'signup' => self::signup($data),
            'forgot' => LostPassword::request((string) ($data['user_login'] ?? '')),
            default  => AuthResult::fail(__('Unknown request.', 'turgor-exam-engine')),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function signup(array $data): AuthResult
    {
        $created = Signup::register($data);

        if (! $created->ok) {
            return $created;
        }

        $user = get_userdata($created->userId);

        if (! $user instanceof \WP_User) {
            return AuthResult::fail(__('We could not create that account.', 'turgor-exam-engine'));
        }

        // Sign in through core's wp_authenticate(), not just our own gate, so
        // an approval or lockout plugin hooked on `authenticate` is honoured
        // (Login::gateAuthenticate still applies turgee_auth_can_login there).
        $signedIn = wp_authenticate($user->user_login, (string) ($data['pass1'] ?? ''));

        // The account exists but may not sign in yet (an add-on is holding it,
        // e.g. for email verification). Say why instead of redirecting.
        if ($signedIn instanceof \WP_Error) {
            return AuthResult::ok(wp_strip_all_tags($signedIn->get_error_message()), '', $user->ID);
        }

        Login::startSession($user, false);

        return AuthResult::ok('', Redirect::target((string) ($data['redirect_to'] ?? ''), $user, 'signup'), $user->ID);
    }
}
