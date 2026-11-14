<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use WP_User;

/**
 * Where a visitor lands after signing in or signing up.
 *
 * The requested address came from a form field or query string, so it is
 * never trusted: wp_validate_redirect() drops anything that is not this
 * site. With no usable address the student goes to the dashboard page
 * (StudentPages) if the site has one, otherwise the home page. Pro's role-based redirects hook
 * turgee_auth_redirect AFTER this validation, so they can only choose among
 * addresses the site itself supplies.
 */
final class Redirect
{
    public static function target(string $requested, ?WP_User $user, string $context): string
    {
        $safe = $requested !== '' ? wp_validate_redirect($requested, '') : '';
        // Blank, the Sign in page itself, or (for a student) wp-admin means
        // "no real preference": StudentPages sends those to the dashboard
        // page when the site has one, and to the home page otherwise.
        $url  = StudentPages::afterLogin($safe, $user);

        $filtered = apply_filters('turgee_auth_redirect', $url, $user, $context);

        // A callback that returns nothing usable (false, '', an array) must
        // not blank the address; keep the validated one.
        return is_string($filtered) && $filtered !== '' ? $filtered : $url;
    }
}
