<?php

declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Admin\Onboarding;
use Turgor\LMS\Content\SignIn;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Render\FrontEndLogin;
use WP_User;

/**
 * The student's own pages and where they land: the My courses page (the
 * "My account" page Setup makes, carrying the profile with their courses
 * first), where signing in and out leads, and an optional My courses /
 * Sign in menu link. Pro's Student Dashboard add-on can take the place of
 * the My courses page through 'turgee_student_home_url'.
 *
 * The rules themselves are in Landing; this class reads the settings and
 * WordPress, and hooks them in:
 *
 *   - Redirect::target() (this plugin's own sign-in page and popup, and Pro's
 *     Google sign-in) asks afterLogin() before the turgee_auth_redirect
 *     filter, so Pro's role-based redirects still have the last word.
 *   - login_redirect covers wp-login.php and login plugins that use it.
 *   - logout_redirect covers every Sign out link built with wp_logout_url().
 *
 * Nothing changes until there is a dashboard page: with none, sign-in lands
 * exactly where it did before.
 */
final class StudentPages
{
    public const DASHBOARD_OPTION    = 'turgee_dashboard_page';
    public const AFTER_LOGIN_OPTION  = 'turgee_after_login';
    public const AFTER_LOGOUT_OPTION = 'turgee_after_logout';
    public const MENU_OPTION         = 'turgee_account_menu_location';

    public static function boot(): void
    {
        add_filter('login_redirect', [self::class, 'loginRedirect'], 20, 3);
        add_filter('logout_redirect', [self::class, 'logoutRedirect'], 20, 3);
        add_filter('wp_nav_menu_items', [self::class, 'menuItems'], 10, 2);
    }

    /**
     * The dashboard page id: the page chosen in Settings, otherwise the
     * "My account" page the setup screen made. 0 when there is neither.
     */
    public static function dashboardPageId(): int
    {
        $chosen = (int) get_option(self::DASHBOARD_OPTION, 0);

        if ($chosen > 0 && get_post_status($chosen) === 'publish') {
            return $chosen;
        }

        $made = (int) (Onboarding::standardPages()['my-account'] ?? 0);

        return $made > 0 && get_post_status($made) === 'publish' ? $made : 0;
    }

    /**
     * The student's home page: where sign-in lands and every "My courses"
     * link points. The free plugin's own My courses page unless a filter on
     * 'turgee_student_home_url' supplies another - Turgor Exam Engine Pro's
     * Student Dashboard add-on does, with the page carrying its dashboard.
     * A filtered address must be on this site; anything else is ignored.
     */
    public static function dashboardUrl(): ?string
    {
        $own = self::ownPageUrl();

        /**
         * Filters the student home page address.
         *
         * @param string|null $url The free plugin's My courses page, or null when there is none.
         */
        $filtered = apply_filters('turgee_student_home_url', $own);

        if (is_string($filtered) && $filtered !== '' && wp_validate_redirect($filtered, '') !== '') {
            return $filtered;
        }

        return $own;
    }

    /** The free plugin's own My courses page, ignoring the filter. */
    public static function ownPageUrl(): ?string
    {
        $id  = self::dashboardPageId();
        $url = $id > 0 ? get_permalink($id) : false;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** The Courses page the setup screen made, if it is still there. */
    public static function coursesUrl(): ?string
    {
        $id  = (int) (Onboarding::standardPages()['courses'] ?? 0);
        $url = $id > 0 && get_post_status($id) === 'publish' ? get_permalink($id) : false;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public static function afterLoginMode(): string
    {
        $mode = (string) get_option(self::AFTER_LOGIN_OPTION, Landing::AFTER_LOGIN_RETURN);

        return in_array($mode, Landing::AFTER_LOGIN_MODES, true) ? $mode : Landing::AFTER_LOGIN_RETURN;
    }

    public static function afterLogoutMode(): string
    {
        $mode = (string) get_option(self::AFTER_LOGOUT_OPTION, Landing::AFTER_LOGOUT_CURRENT);

        return in_array($mode, Landing::AFTER_LOGOUT_MODES, true) ? $mode : Landing::AFTER_LOGOUT_CURRENT;
    }

    public static function menuLocation(): string
    {
        return (string) get_option(self::MENU_OPTION, '');
    }

    /**
     * @throws \InvalidArgumentException For a page that is not a published page.
     */
    public static function save(int $dashboardPage, string $afterLogin, string $afterLogout, string $menuLocation): void
    {
        if ($dashboardPage > 0 && (get_post_type($dashboardPage) !== 'page' || get_post_status($dashboardPage) !== 'publish')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where displayed (esc_html in the admin notice)
            throw new \InvalidArgumentException(__('Choose a published page for the My courses page.', 'turgor-exam-engine'));
        }

        $menus = array_keys((array) get_registered_nav_menus());

        update_option(self::DASHBOARD_OPTION, max(0, $dashboardPage), false);
        update_option(self::AFTER_LOGIN_OPTION, in_array($afterLogin, Landing::AFTER_LOGIN_MODES, true) ? $afterLogin : Landing::AFTER_LOGIN_RETURN, false);
        update_option(self::AFTER_LOGOUT_OPTION, in_array($afterLogout, Landing::AFTER_LOGOUT_MODES, true) ? $afterLogout : Landing::AFTER_LOGOUT_CURRENT, false);
        update_option(self::MENU_OPTION, in_array($menuLocation, $menus, true) ? $menuLocation : '', false);
    }

    /**
     * Where a sign-in should land, given an already-validated address ('' if none).
     */
    public static function afterLogin(string $validated, ?WP_User $user): string
    {
        return Landing::afterLogin(
            $validated,
            self::afterLoginMode(),
            self::dashboardUrl(),
            FrontEndLogin::loginPageUrl(),
            admin_url(),
            home_url('/'),
            $user instanceof WP_User && user_can($user, 'edit_posts')
        );
    }

    /**
     * login_redirect: wp-login.php and login plugins that apply it.
     *
     * @param mixed $redirect
     * @param mixed $requested
     * @param mixed $user
     * @return mixed
     */
    public static function loginRedirect($redirect, $requested = '', $user = null)
    {
        // A failed sign-in passes a WP_Error; leave it alone. So does a site
        // with no dashboard page: nothing here then changes core's choice.
        // Staff keep core's choice (wp-admin, or what they asked for).
        if (! $user instanceof WP_User || self::dashboardUrl() === null || user_can($user, 'edit_posts')) {
            return $redirect;
        }

        $requested = is_string($requested) ? $requested : '';
        $validated = $requested !== '' ? wp_validate_redirect($requested, '') : '';

        return self::afterLogin($validated, $user);
    }

    /**
     * logout_redirect.
     *
     * @param mixed $redirect
     * @param mixed $requested
     * @param mixed $user
     * @return mixed
     */
    public static function logoutRedirect($redirect, $requested = '', $user = null)
    {
        unset($user);

        $requested = is_string($requested) && $requested !== '' ? wp_validate_redirect($requested, '') : '';

        $target = Landing::afterLogout(
            self::afterLogoutMode(),
            $requested,
            $requested !== '' ? self::courseUrlFor($requested) : null,
            home_url('/'),
            SignIn::url('')
        );

        return $target !== '' ? $target : $redirect;
    }

    /**
     * The course page for a lesson, topic or quiz address; null for anything else.
     */
    public static function courseUrlFor(string $url): ?string
    {
        $postId = url_to_postid($url);

        if ($postId <= 0 || ! in_array(get_post_type($postId), array_merge(Types::steps(), [Types::quiz()]), true)) {
            return null;
        }

        $courseId = CourseAccess::courseIdForStep($postId);

        if ($courseId === null || get_post_status($courseId) !== 'publish') {
            return null;
        }

        $link = get_permalink($courseId);

        return is_string($link) ? $link : null;
    }

    /**
     * Adds "My courses" (signed in) or "Sign in" (signed out) to the end of
     * the menu in the location chosen in Settings.
     *
     * @param mixed $items
     * @param mixed $args
     * @return mixed
     */
    public static function menuItems($items, $args = null)
    {
        $location = self::menuLocation();

        if ($location === '' || ! is_string($items) || ! is_object($args) || ($args->theme_location ?? '') !== $location) {
            return $items;
        }

        return $items . self::menuItem();
    }

    public static function menuItem(): string
    {
        if (is_user_logged_in()) {
            $dashboard = self::dashboardUrl();

            if ($dashboard === null) {
                return '';
            }

            return sprintf(
                '<li class="menu-item tg-account-menu-item tg-account-menu-item--in"><a href="%s">%s</a></li>',
                esc_url($dashboard),
                esc_html__('My courses', 'turgor-exam-engine')
            );
        }

        return '<li class="menu-item tg-account-menu-item tg-account-menu-item--out">'
            . SignIn::link(__('Sign in', 'turgor-exam-engine'), LoginButton::currentAddress())
            . '</li>';
    }
}
