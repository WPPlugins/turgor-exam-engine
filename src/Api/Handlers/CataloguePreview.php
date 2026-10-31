<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Brand;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\CourseReader;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/catalogue-preview - the site's public course list, for a
 * preview of how the site would look as an app.
 *
 * OFF UNTIL THE SITE OWNER TURNS IT ON
 *
 * Every other catalogue route needs a signed-in student. This one answers
 * anyone, so it is a setting the owner switches on (Settings → App preview),
 * and while it is off the route says so with a 403 and nothing else.
 *
 * ONLY WHAT THE SITE ALREADY SHOWS THE WORLD
 *
 * Published, non-password-protected courses: title, excerpt, image and lesson
 * count, plus the site's name, icon and brand colour. No lesson text, no
 * prices, no students, no progress - nothing a visitor could not read on the
 * course pages themselves.
 */
final class CataloguePreview
{
    public const OPTION = 'turgee_catalogue_preview';

    /** A preview needs a screenful, not the whole catalogue. */
    public const LIMIT = 50;

    public static function enabled(): bool
    {
        return get_option(self::OPTION) === '1';
    }

    public static function setEnabled(bool $on): void
    {
        update_option(self::OPTION, $on ? '1' : '0', false);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function handle(WP_REST_Request $request)
    {
        if (! self::enabled()) {
            return new WP_Error(
                'turgee_catalogue_preview_off',
                __('This site has not turned on the app preview.', 'turgor-exam-engine'),
                ['status' => 403]
            );
        }

        $courses = get_posts([
            'post_type'        => Types::course(),
            'post_status'      => 'publish',
            'has_password'     => false,
            'posts_per_page'   => self::LIMIT,
            'orderby'          => 'menu_order date',
            'order'            => 'ASC',
            'suppress_filters' => false,
        ]);

        $courseIds = array_map(static fn ($post): int => (int) $post->ID, $courses);
        $lessons   = CourseReader::lessonCounts($courseIds);

        $payload = [];

        foreach ($courses as $post) {
            $courseId = (int) $post->ID;

            $payload[] = [
                'id'            => $courseId,
                // Same decoding as the courses route: this is JSON, not HTML.
                'title'         => html_entity_decode((string) get_the_title($courseId), ENT_QUOTES, 'UTF-8'),
                'excerpt'       => html_entity_decode(wp_strip_all_tags((string) get_the_excerpt($courseId)), ENT_QUOTES, 'UTF-8'),
                'thumbnail_url' => get_the_post_thumbnail_url($courseId, 'large') ?: null,
                'total_lessons' => $lessons[$courseId] ?? 0,
                'url'           => (string) get_permalink($courseId),
            ];
        }

        $response = new WP_REST_Response([
            'site' => [
                'name'        => html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
                'url'         => home_url('/'),
                'icon_url'    => get_site_icon_url(512) ?: null,
                'brand_color' => Brand::color(),
            ],
            'courses' => $payload,
        ], 200);

        // Public and the same for every visitor; a short cache keeps a burst of
        // preview loads off a small host.
        $response->header('Cache-Control', 'public, max-age=300');

        return $response;
    }
}
