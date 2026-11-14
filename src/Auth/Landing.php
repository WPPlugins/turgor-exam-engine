<?php

declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where a student lands after signing in or out - the rules only.
 *
 * Pure PHP on purpose: every WordPress lookup (the options, the page
 * addresses, whether the user is staff) is done by StudentPages and passed
 * in, so the decisions can be unit-tested without WordPress.
 *
 * WHY "THE SIGN IN PAGE ITSELF" COUNTS AS NO PREFERENCE. Someone who opens the
 * Sign in page directly has nowhere to go back to, and the form's return
 * address defaults to the page it is on. Sending them back there showed a
 * page saying "Signed in as ..." and nothing else: a dead end. With a
 * dashboard page set, they go there instead.
 *
 * WHY wp-admin COUNTS AS NO PREFERENCE FOR STUDENTS. wp-login.php sends anyone
 * who did not ask for a page to wp-admin, where a student only has their
 * profile screen. Staff (anyone who can edit posts) keep that behaviour.
 */
final class Landing
{
    public const AFTER_LOGIN_RETURN    = 'return';
    public const AFTER_LOGIN_DASHBOARD = 'dashboard';
    public const AFTER_LOGIN_MODES     = [self::AFTER_LOGIN_RETURN, self::AFTER_LOGIN_DASHBOARD];

    public const AFTER_LOGOUT_CURRENT = 'current';
    public const AFTER_LOGOUT_HOME    = 'home';
    public const AFTER_LOGOUT_SIGN_IN = 'signin';
    public const AFTER_LOGOUT_MODES   = [self::AFTER_LOGOUT_CURRENT, self::AFTER_LOGOUT_HOME, self::AFTER_LOGOUT_SIGN_IN];

    /**
     * @param string      $validated  The requested address, already validated as same-site ('' when none).
     * @param string      $mode       One of AFTER_LOGIN_MODES.
     * @param string|null $dashboard  The student dashboard page, or null when the site has none.
     * @param string|null $signInPage The page carrying the sign-in form, if any.
     * @param string      $adminUrl   admin_url().
     * @param string      $fallback   Where to go when nothing else applies (the home page).
     * @param bool        $isStaff    Whether the user can edit posts.
     */
    public static function afterLogin(
        string $validated,
        string $mode,
        ?string $dashboard,
        ?string $signInPage,
        string $adminUrl,
        string $fallback,
        bool $isStaff
    ): string {
        $requested = $validated !== '' ? $validated : $fallback;

        if ($dashboard === null || $dashboard === '' || $isStaff) {
            return $requested;
        }

        if ($mode === self::AFTER_LOGIN_DASHBOARD) {
            return $dashboard;
        }

        if (
            $validated === ''
            || ($signInPage !== null && self::samePage($validated, $signInPage))
            || self::isUnder($validated, $adminUrl)
        ) {
            return $dashboard;
        }

        return $validated;
    }

    /**
     * @param string      $mode       One of AFTER_LOGOUT_MODES.
     * @param string      $requested  The address the Sign out link asked for ('' when none).
     * @param string|null $courseUrl  The course page, when $requested is a lesson, topic or quiz.
     * @param string      $home       home_url('/').
     * @param string      $signIn     The sign-in address.
     * @return string The address to land on, or '' to leave WordPress's own choice alone.
     */
    public static function afterLogout(string $mode, string $requested, ?string $courseUrl, string $home, string $signIn): string
    {
        if ($mode === self::AFTER_LOGOUT_HOME) {
            return $home;
        }

        if ($mode === self::AFTER_LOGOUT_SIGN_IN) {
            return $signIn;
        }

        // Back where they were - except that a lesson or quiz they could
        // open a moment ago is now a "Please sign in" notice, so its course
        // page (which says how to join) is the better place to be.
        if ($requested === '') {
            return '';
        }

        return $courseUrl !== null && $courseUrl !== '' ? $courseUrl : $requested;
    }

    /**
     * Whether two addresses name the same page: same host and path, ignoring
     * the query string, the fragment and a trailing slash.
     */
    public static function samePage(string $a, string $b): bool
    {
        $pa = self::parts($a);
        $pb = self::parts($b);

        if ($pa === null || $pb === null) {
            return false;
        }

        $hostsAgree = $pa['host'] === '' || $pb['host'] === '' || $pa['host'] === $pb['host'];

        // Plain permalinks (?page_id=5, ?p=7) put every page on the path "/",
        // so the query keys that name a post must agree too. Others, such as
        // redirect_to, do not make it a different page.
        return $hostsAgree && $pa['path'] === $pb['path'] && $pa['id'] === $pb['id'];
    }

    /**
     * Whether $url is $base or a page below it (wp-admin and anything in it).
     */
    public static function isUnder(string $url, string $base): bool
    {
        $pu = self::parts($url);
        $pb = self::parts($base);

        if ($pu === null || $pb === null) {
            return false;
        }

        if ($pu['host'] !== '' && $pb['host'] !== '' && $pu['host'] !== $pb['host']) {
            return false;
        }

        return $pu['path'] === $pb['path'] || str_starts_with($pu['path'] . '/', $pb['path'] . '/');
    }

    /**
     * @return array{host:string, path:string, id:array<string, string>}|null
     */
    private static function parts(string $url): ?array
    {
        $parsed = parse_url($url); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress in the unit suite

        if (! is_array($parsed)) {
            return null;
        }

        $path = rtrim((string) ($parsed['path'] ?? ''), '/');

        $query = [];
        parse_str((string) ($parsed['query'] ?? ''), $query);

        $id = [];

        foreach (['p', 'page_id', 'post_type', 'name', 'pagename', 'attachment_id'] as $key) {
            if (isset($query[$key]) && is_scalar($query[$key]) && (string) $query[$key] !== '') {
                $id[$key] = (string) $query[$key];
            }
        }

        return [
            'host' => strtolower((string) ($parsed['host'] ?? '')),
            'path' => $path === '' ? '/' : $path,
            'id'   => $id,
        ];
    }
}
