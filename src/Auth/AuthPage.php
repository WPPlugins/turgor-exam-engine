<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Handles a login/signup form posted to the `[turgee_login]` page.
 *
 * WHY template_redirect, NOT THE SHORTCODE. A sign-in sets cookies and
 * redirects, and both must happen before the theme prints a byte. The
 * shortcode runs during output, far too late. So the POST is processed here,
 * early; on failure the result is kept for the shortcode to display next to
 * the same form, so the visitor keeps what they were doing.
 */
final class AuthPage
{
    private static ?AuthResult $last = null;
    private static string $lastView  = '';

    public static function boot(): void
    {
        add_action('template_redirect', [self::class, 'handle'], 5);
    }

    public static function handle(): void
    {
        if (strtoupper(sanitize_text_field(wp_unslash((string) ($_SERVER['REQUEST_METHOD'] ?? '')))) !== 'POST') {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- public sign-in forms carry no nonce by design; see AuthScreens
        $redirect = self::process(wp_unslash($_POST));

        if ($redirect !== null) {
            wp_safe_redirect($redirect);
            exit;
        }
    }

    /**
     * @param array<string, mixed> $post Unslashed POST data.
     * @return string|null The address to redirect to, or null to stay on the page.
     */
    public static function process(array $post): ?string
    {
        if (! isset($post['turgee_auth_view'])) {
            return null;
        }

        $view = sanitize_key((string) $post['turgee_auth_view']);

        self::$lastView = $view;
        self::$last     = AuthFlow::submit($view, $post);

        return self::$last->ok && self::$last->redirect !== '' ? self::$last->redirect : null;
    }

    public static function last(): ?AuthResult
    {
        return self::$last;
    }

    public static function lastView(): string
    {
        return self::$lastView;
    }

    public static function reset(): void
    {
        self::$last     = null;
        self::$lastView = '';
    }
}
