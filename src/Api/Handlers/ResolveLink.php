<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\Types;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/resolve-link?url={url} - which course or lesson a website link
 * points at, so the app can open its own screen for it.
 *
 * WHY THE SERVER AND NOT THE APP
 *
 * The app opens a live production site course and lesson links as Android App Links,
 * but everything it navigates by is a post ID, and the URL carries a slug. The
 * slug-to-post mapping lives in the permalink settings, which LearnDash can
 * make nested (/courses/{course}/lessons/{lesson}/) or flat (/lessons/{lesson}/)
 * - PostTypes' own docblock records how badly guessing that has gone before.
 * Asking WordPress means the app never has to know which scheme the site uses.
 *
 * Response: {type: "course" | "lesson", course_id, lesson_id}. lesson_id is
 * null for a course. A topic is reported as a lesson, because the app treats
 * lessons and topics as one flat sequence of steps (see Quizzes).
 *
 * WHAT IT REFUSES
 *
 * Anything that is not a published course, lesson or topic on THIS site 404s.
 * Only published posts are resolved, so the answer is no more than visiting
 * the URL in a browser would reveal - which is why the route needs no login.
 * The app gets the link before it knows whether the student is signed in.
 */
final class ResolveLink
{

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function handle(WP_REST_Request $request)
    {
        $post = self::postFor((string) $request->get_param('url'));

        if ($post === null) {
            return new WP_Error(
                'tg_link_not_found',
                __('That link is not a course or lesson on this site.', 'turgor-exam-engine'),
                ['status' => 404]
            );
        }

        if ($post->post_type === Types::course()) {
            return new WP_REST_Response([
                'type'      => 'course',
                'course_id' => $post->ID,
                'lesson_id' => null,
            ], 200);
        }

        $courseId = CourseAccess::courseIdForUserStep(get_current_user_id(), $post->ID);

        // A step in no course has no screen in the app to open it on.
        if ($courseId === null) {
            return new WP_Error(
                'tg_link_not_found',
                __('That lesson does not belong to a course.', 'turgor-exam-engine'),
                ['status' => 404]
            );
        }

        return new WP_REST_Response([
            'type'      => 'lesson',
            'course_id' => $courseId,
            'lesson_id' => $post->ID,
        ], 200);
    }

    public static function postFor(string $url): ?WP_Post
    {
        $parts = wp_parse_url($url);

        if (! is_array($parts) || ! self::isThisSite($parts['host'] ?? '')) {
            return null;
        }

        $types = array_merge([Types::course()], Types::steps());

        // url_to_postid() reads the site's own rewrite rules, so it is right
        // for whichever permalink scheme is configured.
        $post = get_post(url_to_postid($url)) ?? self::fromQueryVar($parts, $types);

        $path = trim((string) ($parts['path'] ?? ''), '/');

        // A course is only trusted when the link IS the course's own address.
        // LearnDash builds nested step URLs in a post_type_link filter, not
        // the permastruct, and url_to_postid() can land on the course for
        // /courses/{course}/lessons/{lesson}/ - opening the course there
        // would quietly drop the lesson the link was about.
        if ($post instanceof WP_Post && self::isOpenable($post, $types)) {
            $own = trim((string) wp_parse_url((string) get_permalink($post), PHP_URL_PATH), '/');

            if ($post->post_type !== Types::course() || $own === $path || self::namedInQuery($post, $parts)) {
                return $post;
            }
        }

        // The last path segment is still the step's slug.
        $segments = array_values(array_filter(explode('/', $path)));
        $slug     = sanitize_title((string) end($segments));

        if ($slug === '') {
            return null;
        }

        // A post whose own address is the link wins outright. Failing that,
        // the most specific type with that slug: a slug shared by a lesson and
        // its course is far likelier on a nested lesson URL than a course one.
        $fallback = null;

        foreach (array_merge(Types::steps(), [Types::course()]) as $type) {
            $found = get_posts([
                'name'             => $slug,
                'post_type'        => $type,
                'post_status'      => 'publish',
                'posts_per_page'   => 1,
            ]);

            if ($found === []) {
                continue;
            }

            $own = trim((string) wp_parse_url((string) get_permalink($found[0]), PHP_URL_PATH), '/');

            if ($own === $path) {
                return $found[0];
            }

            $fallback ??= $found[0];
        }

        return $fallback;
    }

    /**
     * @param string[] $types
     */
    /**
     * The post a ?{post type}=slug link names. url_to_postid() ignores those
     * once pretty permalinks are on, though WordPress still serves them.
     *
     * @param array<string, mixed> $parts wp_parse_url() of the link
     * @param string[]             $types
     */
    private static function fromQueryVar(array $parts, array $types): ?WP_Post
    {
        parse_str((string) ($parts['query'] ?? ''), $query);

        foreach ($types as $type) {
            $object = get_post_type_object($type);
            $var    = $object !== null && is_string($object->query_var) ? $object->query_var : '';

            if ($var === '' || ! isset($query[$var]) || ! is_string($query[$var])) {
                continue;
            }

            $post = get_page_by_path(sanitize_title($query[$var]), OBJECT, $type);

            if ($post instanceof WP_Post) {
                return $post;
            }
        }

        return null;
    }

    /**
     * Whether a plain link names this post itself: ?p=22, or ?{post type}=slug.
     *
     * Those links have no path to compare with the course's own address, and
     * there is no nested lesson in them to drop, so the course is the answer.
     *
     * @param array<string, mixed> $parts wp_parse_url() of the link
     */
    private static function namedInQuery(WP_Post $post, array $parts): bool
    {
        if (trim((string) ($parts['path'] ?? ''), '/') !== trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/')) {
            return false;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);

        if (isset($query['p']) && absint($query['p']) === (int) $post->ID) {
            return true;
        }

        $type = get_post_type_object($post->post_type);
        $var  = $type !== null && is_string($type->query_var) ? $type->query_var : '';

        return $var !== '' && isset($query[$var]) && sanitize_title((string) $query[$var]) === $post->post_name;
    }

    private static function isOpenable(WP_Post $post, array $types): bool
    {
        return $post->post_status === 'publish' && in_array($post->post_type, $types, true);
    }

    /**
     * The site's own host, with or without a leading www.
     */
    private static function isThisSite(string $host): bool
    {
        $strip = static fn (string $h): string => preg_replace('/^www\./', '', strtolower($h)) ?? '';
        $home  = (string) wp_parse_url(home_url(), PHP_URL_HOST);

        return $host !== '' && $strip($host) === $strip($home);
    }
}
