<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\SignIn;

/**
 * `[turgee_login_button]` - a Sign in (or Create account) button a site owner
 * can drop into a page, a widget area or an Elementor/Gutenberg block.
 *
 * ONE LINK, TWO BEHAVIOURS. It is a real link to the site's sign-in address
 * (SignIn::url(), so a custom address or the [turgee_login] page is honoured
 * and it works without JavaScript) that also carries the popup trigger class
 * when the popup is on, so a click opens the popup instead. When the site has
 * set its own sign-in address the trigger class is left off - another login
 * plugin owns that experience - and this is just a link to it.
 *
 * SIGNED-IN VISITORS get a Sign out link instead (turn it off with
 * logout="no"), so one shortcode in a header works for both states.
 */
final class LoginButton
{
    public const TAG = 'turgee_login_button';

    public static function boot(): void
    {
        add_shortcode(self::TAG, [self::class, 'render']);
    }

    /**
     * @param array<string, mixed>|string $atts
     */
    public static function render($atts = []): string
    {
        $atts = shortcode_atts([
            'label'        => '',
            'view'         => 'login',
            'class'        => '',
            'redirect'     => '',
            'logout'       => 'yes',
            'logout_label' => '',
            'account'      => 'no',
            'account_label' => '',
        ], is_array($atts) ? $atts : [], self::TAG);

        $returnTo = (string) $atts['redirect'] !== '' ? esc_url_raw((string) $atts['redirect']) : self::currentAddress();
        $returnTo = $returnTo !== '' ? $returnTo : home_url('/');
        $classes  = trim('tg-login-button ' . self::classes((string) $atts['class']));

        if (is_user_logged_in()) {
            if (in_array(strtolower(trim((string) $atts['logout'])), ['no', 'false', '0'], true)) {
                return '';
            }

            $label = (string) $atts['logout_label'] !== '' ? (string) $atts['logout_label'] : __('Sign out', 'turgor-exam-engine');

            $signOut = sprintf(
                '<a class="%s" href="%s">%s</a>',
                esc_attr($classes . ' tg-login-button--out'),
                esc_url(wp_logout_url($returnTo)),
                esc_html($label)
            );

            return self::accountLink($atts, $classes) . $signOut;
        }

        $view = strtolower(trim((string) $atts['view'])) === 'signup' && Signup::enabled() ? 'signup' : 'login';
        $href = SignIn::url($returnTo);

        if ($view === 'signup') {
            $href = add_query_arg('turgee_action', 'signup', $href);
        }

        if (Auth::popupEnabled()) {
            $classes .= ' tg-auth-open';
        }

        $label = (string) $atts['label'] !== ''
            ? (string) $atts['label']
            : ($view === 'signup' ? __('Create account', 'turgor-exam-engine') : __('Sign in', 'turgor-exam-engine'));

        return sprintf(
            '<a class="%s" href="%s" data-tg-auth-view="%s">%s</a>',
            esc_attr($classes),
            esc_url($href),
            esc_attr($view),
            esc_html($label)
        );
    }

    /**
     * account="yes": a "My courses" link to the student home page in
     * front of Sign out, so one shortcode in a header gives a signed-in
     * student the way back to their courses. Nothing when the site has no
     * My courses page.
     *
     * @param array<string, mixed> $atts
     */
    private static function accountLink(array $atts, string $classes): string
    {
        if (! in_array(strtolower(trim((string) $atts['account'])), ['yes', 'true', '1'], true)) {
            return '';
        }

        $dashboard = StudentPages::dashboardUrl();

        if ($dashboard === null) {
            return '';
        }

        $label = (string) $atts['account_label'] !== '' ? (string) $atts['account_label'] : __('My courses', 'turgor-exam-engine');

        return sprintf(
            '<a class="%s" href="%s">%s</a> ',
            esc_attr($classes . ' tg-login-button--account'),
            esc_url($dashboard),
            esc_html($label)
        );
    }

    /**
     * Where to come back to. get_permalink() is only right on a single post
     * or page; in a header, an archive or a search it names whatever post the
     * loop last touched, so there the address being viewed is used instead.
     * It is rebuilt from the home origin plus the request path, so a host or
     * scheme smuggled into REQUEST_URI cannot leave the site.
     */
    public static function currentAddress(): string
    {
        if (is_singular()) {
            return (string) get_permalink();
        }

        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash((string) $_SERVER['REQUEST_URI']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- escaped by esc_url_raw() below, which keeps valid percent-encoding

        if ($uri === '' || $uri[0] !== '/' || str_starts_with($uri, '//')) {
            return home_url('/');
        }

        $home   = wp_parse_url(home_url('/'));
        $origin = ($home['scheme'] ?? 'http') . '://' . ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');

        return esc_url_raw($origin . $uri);
    }

    private static function classes(string $classes): string
    {
        $parts = preg_split('/\s+/', trim(html_entity_decode($classes, ENT_QUOTES))) ?: [];

        return implode(' ', array_unique(array_filter(array_map('sanitize_html_class', $parts))));
    }
}
