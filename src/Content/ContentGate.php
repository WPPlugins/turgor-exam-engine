<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;

/**
 * Keeps a lesson's body out of every place except the page that checks access.
 *
 * LessonPage swaps the body for a lock notice, but only on the lesson's own
 * page (the main query of a singular view). The same post is also served by
 * the core REST API (`/wp/v2/<lesson type>`), by the feeds, and as the
 * auto-made excerpt on search and archive pages, and none of those go through
 * that check. Lessons are public post types with REST switched on - the block
 * editor needs that - so without this a signed-out visitor could read a paid
 * lesson from /wp-json.
 *
 * Two filters cover it. `the_content` at priority 1 empties the body of a step
 * the reader may not open, wherever it is asked for. `get_the_excerpt` does
 * the same for a generated excerpt; an excerpt a person wrote by hand is a
 * teaser on purpose and is left alone.
 *
 * Not applied to the lesson's own page (LessonPage shows its notice there),
 * to anyone who may edit the post, or while LearnDash is serving the lessons.
 */
final class ContentGate
{
    public static function boot(): void
    {
        add_filter('the_content', [self::class, 'gateContent'], 1);
        add_filter('get_the_excerpt', [self::class, 'gateExcerpt'], 99, 2);
    }

    public static function gateContent(string $content): string
    {
        // The step's own page: LessonPage draws the lock notice there.
        if (is_singular(Types::steps()) && in_the_loop() && is_main_query()) {
            return $content;
        }

        $postId = (int) get_the_ID();

        return self::blocked($postId) ? '' : $content;
    }

    /**
     * @param mixed $post
     */
    public static function gateExcerpt(string $excerpt, $post = null): string
    {
        $post = get_post($post);

        if (! $post instanceof \WP_Post || trim((string) $post->post_excerpt) !== '') {
            return $excerpt;
        }

        return self::blocked((int) $post->ID) ? '' : $excerpt;
    }

    /**
     * Whether this post is a lesson or sub-lesson the current reader may not open.
     */
    public static function blocked(int $postId): bool
    {
        if ($postId <= 0 || ! in_array(get_post_type($postId), Types::steps(), true)) {
            return false;
        }

        if (LessonPage::learnDashIsRendering()) {
            return false;
        }

        if (current_user_can('edit_post', $postId)) {
            return false;
        }

        return ! CourseAccess::userCanReadStep(get_current_user_id(), $postId);
    }
}
