<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A small per-IP, per-action attempt counter kept in transients - the basic
 * brute-force brake. Pro's Login add-on adds real lockouts; this only stops
 * a script from hammering the forms.
 *
 * The address is REMOTE_ADDR as PHP sees it. Behind a proxy that is the
 * proxy's address, which makes the limit shared; a site in that position can
 * raise it with the turgee_auth_rate_limit filter. Forwarded-for headers are
 * deliberately not trusted: they are client-controlled.
 *
 * FIXED WINDOW. The first recorded attempt starts the window; it does not
 * slide, so a steady trickle cannot keep someone locked out forever.
 */
final class RateLimiter
{
    private const DEFAULT_MAX    = 10;
    private const DEFAULT_WINDOW = 900;

    /**
     * Actions that need a different allowance. 'login_user' counts failures
     * against one account from anywhere, so it is looser than the per-address
     * limit (a stranger can otherwise lock someone out too easily);
     * 'signup_made' counts accounts actually created, which a school or
     * coaching centre behind one address will do in numbers.
     *
     * @var array<string, array{max:int, window:int}>
     */
    private const DEFAULTS = [
        'login_user'  => ['max' => 20, 'window' => 900],
        'signup_made' => ['max' => 30, 'window' => 3600],
    ];

    /**
     * @param string $subject Something besides the visitor's address to count
     *                        against - an account name, so a password can be
     *                        guessed only so often whatever address it comes from.
     */
    public static function tooMany(string $action, string $subject = ''): bool
    {
        $limits = self::limits($action);

        if ($limits['max'] === 0) {
            return false;
        }

        $data = self::read($action, $subject);

        return $data !== null && $data['n'] >= $limits['max'];
    }

    public static function record(string $action, string $subject = ''): void
    {
        $limits = self::limits($action);

        // Switched off: nothing is counted, so nothing is written.
        if ($limits['max'] === 0) {
            return;
        }

        $now    = time();
        $data   = self::read($action, $subject) ?? ['n' => 0, 'until' => $now + $limits['window']];

        $data['n']++;

        set_transient(self::key($action, $subject), $data, max(1, $data['until'] - $now));
    }

    public static function forget(string $action, string $subject = ''): void
    {
        delete_transient(self::key($action, $subject));
    }

    /**
     * @return array{max:int, window:int}
     */
    private static function limits(string $action): array
    {
        $defaults = self::DEFAULTS[$action] ?? ['max' => self::DEFAULT_MAX, 'window' => self::DEFAULT_WINDOW];

        $limits = apply_filters('turgee_auth_rate_limit', $defaults, $action);

        $limits = is_array($limits) ? $limits : [];

        return [
            'max'    => max(0, (int) ($limits['max'] ?? $defaults['max'])),
            'window' => max(60, (int) ($limits['window'] ?? $defaults['window'])),
        ];
    }

    /**
     * @return array{n:int, until:int}|null
     */
    private static function read(string $action, string $subject = ''): ?array
    {
        $data = get_transient(self::key($action, $subject));

        if (! is_array($data) || ! isset($data['n'], $data['until']) || (int) $data['until'] <= time()) {
            return null;
        }

        return ['n' => (int) $data['n'], 'until' => (int) $data['until']];
    }

    /**
     * Counted against the account when there is a subject, whatever address it
     * comes from; against the visitor's address otherwise.
     */
    private static function key(string $action, string $subject = ''): string
    {
        $who = $subject !== '' ? 'u:' . strtolower($subject) : self::clientIp();

        return 'turgee_auth_' . md5($action . '|' . $who);
    }

    /**
     * The visitor's address. REMOTE_ADDR is the only one that cannot be
     * forged, but behind Cloudflare or another proxy it is the proxy's, which
     * would put every visitor in one bucket. A site behind a proxy it trusts
     * returns the real address from this filter, for example:
     *
     *     add_filter('turgee_auth_client_ip', fn ($ip) => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip);
     */
    private static function clientIp(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';

        $filtered = apply_filters('turgee_auth_client_ip', $ip);

        return is_string($filtered) ? sanitize_text_field($filtered) : $ip;
    }
}
