<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Auth\Auth;
use Turgor\LMS\Render\FrontEndLogin;

/**
 * Where every "Sign in" link Turgor draws goes - the course page's free
 * enrol prompt, a locked lesson, a quiz, the profile and dashboard blocks.
 *
 * WHY NOT JUST wp_login_url()
 *
 * Turgor ships a basic login of its own (see Auth\ and Render\FrontEndLogin)
 * and uses it by default; a site that sets a Sign-in page address below keeps
 * whatever login system it already has.
 *
 * A site may sign people in through a popup plugin, a Google/social login,
 * a membership plugin's page, or its own form - and a Sign in button that
 * always lands on wp-login.php is a dead end on all of them. Some of those
 * plugins filter 'login_url' themselves (then nothing here is needed);
 * many do not. When one does, Turgor detects it (externalLoginDetected())
 * and leaves that address and its own popup alone.
 *
 * TWO SETTINGS, TWO FILTERS
 *
 *   - Sign-in page URL (option turgee_sign_in_url): blank uses the Turgor
 *     login page (the page carrying [turgee_login]) if one exists, otherwise
 *     wp_login_url().
 *     `{return}` in it is replaced with the page to come back to (URL-
 *     encoded); without it, `redirect_to=<page>` is appended - the argument
 *     wp-login.php and most login plugins read.
 *   - Extra CSS class (option turgee_sign_in_class): added to every Sign in
 *     link, for login plugins that open a popup from any element carrying
 *     their trigger class. The link's href stays a working fallback.
 *
 * Filters 'turgee_lms_sign_in_url' ($url, $returnTo) and 'turgee_lms_sign_in_class'
 * ($class) let a site decide in code instead; this class registers the
 * settings-backed defaults on them at an early priority, so a site's own
 * callback at the default priority wins. Turgor Exam Engine Pro builds its Sign in
 * links through the same two filters, so it needs no newer core to run -
 * with an older core it simply gets wp_login_url() and no class.
 */
final class SignIn
{
    public const URL_OPTION   = 'turgee_sign_in_url';
    public const CLASS_OPTION = 'turgee_sign_in_class';

    public static function boot(): void
    {
        add_filter('turgee_lms_sign_in_url', [self::class, 'filterUrl'], 5, 2);
        add_filter('turgee_lms_sign_in_class', [self::class, 'filterClass'], 5, 1);
    }

    /**
     * The sign-in URL for a visitor who should come back to $returnTo.
     */
    public static function url(string $returnTo): string
    {
        return (string) apply_filters('turgee_lms_sign_in_url', wp_login_url($returnTo), $returnTo);
    }

    /**
     * Extra class(es) for a Sign in link - already sanitised, space-separated.
     */
    public static function extraClass(): string
    {
        return self::sanitizeClasses((string) apply_filters('turgee_lms_sign_in_class', ''));
    }

    /**
     * A complete Sign in link. $class is the element's own class, which the
     * configured extra class is appended to.
     */
    public static function link(string $label, string $returnTo, string $class = ''): string
    {
        $classes = trim($class . ' ' . self::extraClass());

        return sprintf(
            '<a%s href="%s">%s</a>',
            $classes !== '' ? ' class="' . esc_attr($classes) . '"' : '',
            esc_url(self::url($returnTo)),
            esc_html($label)
        );
    }

    /**
     * @param mixed $url
     * @param mixed $returnTo
     */
    public static function filterUrl($url, $returnTo = ''): string
    {
        $configured = trim((string) get_option(self::URL_OPTION, ''));
        $returnTo   = (string) $returnTo;

        if ($configured === '') {
            // Another plugin already filters login_url: that is the site's
            // sign-in, so it is neither outranked by our page nor given a popup.
            if (self::externalLoginDetected()) {
                return (string) $url;
            }

            // No custom address: prefer the page that carries [turgee_login]
            // over wp-login.php, so the visitor stays inside the site's design.
            $page = FrontEndLogin::loginPageUrl();

            if ($page === null) {
                return (string) $url;
            }

            return $returnTo === '' ? $page : add_query_arg('redirect_to', rawurlencode($returnTo), $page);
        }

        if (str_contains($configured, '{return}')) {
            return str_replace('{return}', rawurlencode($returnTo), $configured);
        }

        return $returnTo === '' ? $configured : add_query_arg('redirect_to', rawurlencode($returnTo), $configured);
    }

    /**
     * @param mixed $class
     */
    public static function filterClass($class): string
    {
        // The popup trigger, unless the site sends Sign in to its own login
        // system - see Auth\Auth::popupEnabled().
        $popup = Auth::popupEnabled() ? 'tg-auth-open' : '';

        return trim((string) $class . ' ' . $popup . ' ' . (string) get_option(self::CLASS_OPTION, ''));
    }

    /**
     * True when some other plugin filters `login_url` (a popup, social or
     * membership login), i.e. wp_login_url() is not core's own address.
     * Turgor's own filters are on turgee_lms_sign_in_url, never login_url, so
     * they cannot make this true.
     */
    public static function externalLoginDetected(): bool
    {
        return wp_login_url() !== site_url('wp-login.php', 'login');
    }

    public static function configuredUrl(): string
    {
        return (string) get_option(self::URL_OPTION, '');
    }

    public static function configuredClass(): string
    {
        return (string) get_option(self::CLASS_OPTION, '');
    }

    /**
     * Saves both settings. The URL must be a same-site or absolute http(s)
     * URL (the `{return}` placeholder survives); anything else is refused
     * rather than stored, since it would be printed into every Sign in link.
     */
    public static function save(string $url, string $class): void
    {
        $url = trim($url);

        if ($url !== '') {
            $check = str_replace('{return}', 'x', $url);

            if (! preg_match('#^(https?://|/)#i', $check) || esc_url_raw($check) === '') {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new \InvalidArgumentException(__('The sign-in page must be a web address starting with https://, http:// or /.', 'turgor-exam-engine'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }

        update_option(self::URL_OPTION, $url, false);
        update_option(self::CLASS_OPTION, self::sanitizeClasses($class), false);
    }

    private static function sanitizeClasses(string $classes): string
    {
        $parts = preg_split('/\s+/', trim($classes)) ?: [];
        $parts = array_filter(array_map('sanitize_html_class', $parts));

        return implode(' ', array_unique($parts));
    }
}
