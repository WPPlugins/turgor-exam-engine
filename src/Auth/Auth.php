<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\SignIn;

/**
 * Wires the auth system. Called once from the plugin bootstrap.
 */
final class Auth
{
    public static function boot(): void
    {
        Login::boot();
        AuthPage::boot();
        LoginButton::boot();
        AuthRest::boot();
        AuthAssets::boot();
        StudentPages::boot();
    }

    /**
     * Whether Sign in links open the popup. Off when the site has pointed
     * Sign in at its own login system (a custom address, or another plugin
     * filtering login_url), so that login is never hijacked; a site can still
     * force either way.
     */
    public static function popupEnabled(): bool
    {
        return (bool) apply_filters('turgee_auth_popup_enabled', SignIn::configuredUrl() === '' && ! SignIn::externalLoginDetected());
    }
}
