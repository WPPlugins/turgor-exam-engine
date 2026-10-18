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

    public static function tooMany(string $action): bool
    {
        $limits = self::limits($action);

        if ($limits['max'] === 0) {
            return false;
        }

        $data = self::read($action);

        return $data !== null && $data['n'] >= $limits['max'];
    }

    public static function record(string $action): void
    {
        $limits = self::limits($action);

        // Switched off: nothing is counted, so nothing is written.
        if ($limits['max'] === 0) {
            return;
        }

        $now    = time();
        $data   = self::read($action) ?? ['n' => 0, 'until' => $now + $limits['window']];

        $data['n']++;

        set_transient(self::key($action), $data, max(1, $data['until'] - $now));
    }

    public static function forget(string $action): void
    {
        delete_transient(self::key($action));
    }

    /**
     * @return array{max:int, window:int}
     */
    private static function limits(string $action): array
    {
        $limits = apply_filters(
            'turgee_auth_rate_limit',
            ['max' => self::DEFAULT_MAX, 'window' => self::DEFAULT_WINDOW],
            $action
        );

        $limits = is_array($limits) ? $limits : [];

        return [
            'max'    => max(0, (int) ($limits['max'] ?? self::DEFAULT_MAX)),
            'window' => max(60, (int) ($limits['window'] ?? self::DEFAULT_WINDOW)),
        ];
    }

    /**
     * @return array{n:int, until:int}|null
     */
    private static function read(string $action): ?array
    {
        $data = get_transient(self::key($action));

        if (! is_array($data) || ! isset($data['n'], $data['until']) || (int) $data['until'] <= time()) {
            return null;
        }

        return ['n' => (int) $data['n'], 'until' => (int) $data['until']];
    }

    private static function key(string $action): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';

        return 'turgee_auth_' . md5($action . '|' . $ip);
    }
}
