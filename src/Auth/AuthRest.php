<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Routes;
use Turgor\LMS\Render\FrontEndLogin;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The popup's two endpoints: fetch a form, post a form.
 *
 * PUBLIC ON PURPOSE. These are sign-in endpoints; a visitor who is not signed
 * in has to be able to call them. They carry no nonce for the reason given in
 * AuthScreens, and are protected by the rate limiter and core's credential
 * checks. Cookies set by a successful submit ride on this response.
 */
final class AuthRest
{
    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register']);
    }

    public static function register(): void
    {
        register_rest_route(Routes::NAMESPACE, '/auth/screen', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'screen'],
            'permission_callback' => '__return_true',
            'args'                => [
                'view'   => ['type' => 'string', 'default' => 'login', 'sanitize_callback' => 'sanitize_key'],
                'return' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'esc_url_raw'],
            ],
        ]);

        register_rest_route(Routes::NAMESPACE, '/auth/submit', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'submit'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function screen(WP_REST_Request $request): WP_REST_Response
    {
        $view = (string) $request->get_param('view');

        if (! in_array($view, AuthFlow::VIEWS, true) || ($view === 'signup' && ! Signup::enabled())) {
            $view = 'login';
        }

        $base = FrontEndLogin::loginPageUrl() ?? wp_login_url();
        $html = AuthScreens::render($view, (string) $request->get_param('return'), null, $base);

        $response = new WP_REST_Response(['view' => $view, 'html' => $html]);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * The popup shows messages with textContent, so tags are stripped and
     * entities (&rsquo; from a translation or core) are decoded to characters.
     */
    private static function plain(string $message): string
    {
        // html_entity_decode, not wp_specialchars_decode: the latter leaves
        // named entities such as &rsquo; alone, which is the case that shows
        // up literally. Decoding after stripping tags is safe because the
        // popup inserts the text with textContent, never as HTML.
        return html_entity_decode(wp_strip_all_tags($message), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function submit(WP_REST_Request $request): WP_REST_Response
    {
        $data   = $request->get_body_params();
        $view   = sanitize_key((string) ($data['turgee_auth_view'] ?? ''));
        $result = AuthFlow::submit($view, $data);

        $response = new WP_REST_Response(
            ['ok' => $result->ok, 'message' => self::plain($result->message), 'redirect' => $result->redirect],
            $result->ok ? 200 : 400
        );
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
