<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Opens the LMS dashboard automatically the first time this plugin is
 * activated - the site owner: "build this page main plugin page which opens after
 * install."
 *
 * WHY A FLAG-AND-REDIRECT RATHER THAN REDIRECTING FROM THE ACTIVATION HOOK
 * ITSELF
 *
 * register_activation_hook() runs before WordPress has finished the
 * activation request - headers may already be sent, and a bulk activation
 * runs it once per plugin selected, not once per page load. The standard
 * pattern (WooCommerce, Elementor and most major plugins use it) is to set
 * a flag during activation and act on it on the VERY NEXT admin_init,
 * which is a normal, redirectable request.
 *
 * NEVER FIRES FOR A BULK ACTIVATION
 *
 * `activate-multi` is WordPress's own marker for "more than one plugin was
 * just turned on from the list screen" - hijacking that request away to
 * this plugin's own dashboard would strand whoever was activating five
 * plugins at once on the wrong screen after the first one.
 *
 * AN AJAX OR WP-CLI REQUEST NEVER CONSUMES THE FLAG
 *
 * admin_init fires on admin-ajax.php too, and a real site running more
 * than a couple of plugins almost always has one firing within seconds of
 * activation on its own - Heartbeat, a dashboard widget's polling, a
 * security or backup plugin's own admin-ajax check-in. That request wins
 * the race to be the first admin_init after activation far more often
 * than the admin's own next click does, so it must not be allowed to
 * consume the flag - see the early return in maybeRedirect() below, added
 * after exactly this happened on a site with several other active
 * plugins. WP-CLI gets the same treatment for the same reason: activating
 * from the command line still runs this file's top-level code on every
 * subsequent request, including whatever a `wp cron event run` or similar
 * fires next.
 *
 * A USER WHO CANNOT MANAGE THE PLUGIN STILL CONSUMES IT
 *
 * That is a real page load, not a race - a flag left standing would fire
 * on some LATER, unrelated admin_init instead, which would be a redirect
 * nobody watching at that moment asked for.
 *
 * BULK ACTIVATION IS CHECKED AT MARK TIME, NOT REDIRECT TIME
 *
 * `activate-multi` is WordPress's own marker for "more than one plugin was
 * just turned on from the list screen," and it is present in the SAME
 * request register_activation_hook() runs in. Checking it here means a
 * bulk activation never sets the flag at all, rather than setting it and
 * hoping something downstream remembers to skip it.
 */
final class ActivationRedirect
{
    public const OPTION = 'turgee_lms_activation_redirect';

    /**
     * The activation hook callback.
     */
    public static function markForRedirect(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading WordPress core's own bulk-activation marker, not processing a form
        if (isset($_GET['activate-multi'])) {
            return;
        }

        add_option(self::OPTION, true, '', false);
    }

    public static function boot(): void
    {
        add_action('admin_init', [self::class, 'maybeRedirect']);
    }

    public static function maybeRedirect(): void
    {
        // Stored as true, read back from the database as "1".
        if (! get_option(self::OPTION)) {
            return;
        }

        // Must return WITHOUT consuming the flag - see the class docblock.
        // This is the one context check that runs before delete_option();
        // every other reason not to redirect (wrong capability) is a real
        // page load and does consume it, in shouldRedirect() below.
        if (wp_doing_ajax() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }

        // Consumed unconditionally from here on - see the class docblock
        // for why a flag that fails the capability check below must not
        // survive to fire on a later, unrelated request.
        delete_option(self::OPTION);

        if (! self::shouldRedirect()) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=' . Menu::SLUG));

        exit;
    }

    /**
     * The capability check, pulled out on its own so it can be tested
     * without the exit() a real redirect requires - the same split this
     * plugin's other admin-post.php handlers use for the identical reason.
     * The ajax/WP-CLI check lives in maybeRedirect() instead, not here,
     * because that one must run BEFORE the flag is consumed - see the
     * class docblock. Deliberately does not look at the flag itself; that
     * is maybeRedirect()'s job, since checking and consuming it belong
     * together.
     */
    public static function shouldRedirect(): bool
    {
        return current_user_can(Menu::CAPABILITY);
    }
}
