<?php
declare(strict_types=1);

namespace Turgor\LMS\Api;

if (! defined('ABSPATH')) {
    exit;
}

use WP_REST_Request;
use WP_REST_Response;

/**
 * The seam the lb/v1 rewrite is delivered through.
 *
 * WHY INTERCEPTION RATHER THAN ROUTE REGISTRATION
 *
 * The endpoints already exist, in lb-app-api.php on the live site - a file
 * that is in no repository and is edited over cPanel. Registering competing
 * routes would collide with it; editing it would mean hand-patching
 * unversioned code on a production host.
 *
 * Neither is necessary. WordPress runs every REST response through
 * `rest_post_dispatch`, so this class can observe the legacy response, compute
 * its own, and decide which one is returned - without the legacy file knowing
 * it exists. Deactivating the plugin is a complete rollback and needs no
 * deploy. That property is the entire reason a per-endpoint cutover against an
 * installed mobile app is safe, so it is the first thing built and the last
 * thing to be compromised.
 *
 * THE JOB IS MOSTLY RESTRAINT
 *
 * Every REST request on the site passes through here, including ones belonging
 * to WordPress core and to other plugins. Anything not explicitly claimed is
 * returned by identity - the same object, not an equal one.
 */
final class Gate
{
    public const MODE_OFF    = 'off';
    public const MODE_SHADOW = 'shadow';
    public const MODE_ON     = 'on';

    /** @var array<int, array{name:string, method:string, pattern:string, handler:callable}> */
    private array $routes;

    /**
     * @param array<int, array{name:string, method:string, pattern:string, handler:callable}> $routes
     */
    public function __construct(array $routes)
    {
        $this->routes = $routes;
    }

    public static function register(): void
    {
        $handlers = self::defaultHandlers();

        // With nothing to serve there is nothing to intercept, and a filter
        // on rest_post_dispatch runs for every REST response on the site -
        // WordPress's own and every other plugin's included.
        if ($handlers === []) {
            return;
        }

        $gate = new self($handlers);

        add_filter('rest_post_dispatch', [$gate, 'filter'], 10, 3);
    }

    /**
     * Deliberately empty. Task 3 builds the seam; Tasks 5 onward fill it.
     *
     * A handler listed here before its own task has run would be one flag away
     * from production, and the flag defaults to off - so an empty default makes
     * shipping unproven code take two mistakes rather than one. A test asserts
     * this stays empty until a handler is genuinely finished.
     *
     * @return array<int, array{name:string, method:string, pattern:string, handler:callable}>
     */
    public static function defaultHandlers(): array
    {
        return [];
    }

    /**
     * @param mixed $result  Usually a WP_REST_Response; can be a WP_Error.
     * @param mixed $server  WP_REST_Server. Unused, part of the hook signature.
     * @return mixed
     */
    public function filter($result, $server, $request)
    {
        if (! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request) {
            return $result;
        }

        // An expired token produced a 401; a missing lesson produced a 404.
        // Serving fresh data over the top of either would turn a refusal into
        // a successful read. Only a response the legacy code considered
        // successful is a candidate for replacement.
        if ($result->get_status() !== 200) {
            return $result;
        }

        $route = $this->match($request);

        if ($route === null) {
            return $result;
        }

        $mode = self::mode($route['name']);

        if ($mode === self::MODE_OFF) {
            return $result;
        }

        try {
            $data = ($route['handler'])($request);
        } catch (\Throwable $e) {
            /**
             * Fires when a new-implementation handler throws.
             *
             * The legacy response is served regardless: a bug in new code
             * degrades to the old behaviour rather than becoming a 500 on a
             * student's phone. This is the only signal that it happened, so
             * something should be listening in production.
             *
             * @param string     $name   Route name.
             * @param \Throwable $e      The exception.
             * @param int        $userId Current user ID, 0 when logged out.
             */
            do_action('turgee_api_handler_failed', $route['name'], $e, get_current_user_id());

            return $result;
        }

        if ($mode === self::MODE_SHADOW) {
            // Both sides computed, legacy served. Task 4 compares them here.
            return $result;
        }

        return new WP_REST_Response($data, $result->get_status(), $result->get_headers());
    }

    /**
     * @return null|array{name:string, method:string, pattern:string, handler:callable}
     */
    private function match(WP_REST_Request $request): ?array
    {
        $method = strtoupper($request->get_method());
        $route  = $request->get_route();

        foreach ($this->routes as $candidate) {
            if ($candidate['method'] === $method && preg_match($candidate['pattern'], $route) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolves the cutover mode for one route.
     *
     * The design named this filter as returning a bool, and that still works:
     * true is `on`, false is `off`. The three-way form adds `shadow`, where
     * both implementations run and the legacy one is served - which is how a
     * cutover gets proven before it is trusted.
     *
     * Anything unrecognised resolves to `off`. A typo in a flag must not serve
     * unproven code, the same fail-safe direction as turgee_course_access
     * defaulting to restricted.
     */
    public static function mode(string $routeName): string
    {
        /**
         * Filters whether an lb/v1 route is served from the new tables.
         *
         * @param bool|string $mode      false/`off`, `shadow`, or true/`on`.
         * @param string      $routeName The route's name, e.g. `courses`.
         */
        $mode = apply_filters('turgee_api_use_new_tables', false, $routeName);

        if ($mode === true) {
            return self::MODE_ON;
        }

        if ($mode === false) {
            return self::MODE_OFF;
        }

        if (is_string($mode) && in_array($mode, [self::MODE_OFF, self::MODE_SHADOW, self::MODE_ON], true)) {
            return $mode;
        }

        return self::MODE_OFF;
    }
}
