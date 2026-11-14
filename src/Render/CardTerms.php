<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use WP_Post;
use WP_Term;

/**
 * The categories a catalog card belongs to, as a hook for the site's own CSS.
 *
 * A catalog that mixes several exams or subjects reads better when each one
 * keeps its own look on every page. Colouring cards by their position in the
 * list cannot do that - the same course moves when another is added - so each
 * card carries the slugs of its terms instead:
 *
 *   <li class="tg-catalog__card" data-terms="biology csir-net">
 *
 * and a site styles them with  .tg-catalog__card[data-terms~="csir-net"] .
 * The plugin itself adds no colours for them.
 *
 * Every public taxonomy on the post counts (course categories and tags,
 * whatever names a site's import gave them). `turgee_lms_catalog_card_terms`
 * lets a site narrow or extend the list.
 */
final class CardTerms
{
    /**
     * The ` data-terms="..."` attribute, with its leading space, or '' when
     * the post has no terms.
     */
    public static function attribute(WP_Post $post): string
    {
        $slugs = self::slugs($post);

        return $slugs === [] ? '' : ' data-terms="' . esc_attr(implode(' ', $slugs)) . '"';
    }

    /**
     * @return string[] Unique, sanitised term slugs, in a stable order.
     */
    public static function slugs(WP_Post $post): array
    {
        $slugs = [];

        foreach (get_object_taxonomies($post, 'objects') as $taxonomy) {
            if (! $taxonomy->public) {
                continue;
            }

            $terms = get_the_terms($post, $taxonomy->name);

            if (! is_array($terms)) {
                continue;
            }

            foreach ($terms as $term) {
                if ($term instanceof WP_Term) {
                    $slugs[] = $term->slug;
                }
            }
        }

        /**
         * Filters the term slugs printed on a catalog card.
         *
         * @param string[] $slugs The card's term slugs.
         * @param WP_Post  $post  The course or quiz the card shows.
         */
        $slugs = (array) apply_filters('turgee_lms_catalog_card_terms', $slugs, $post);

        $clean = [];

        foreach ($slugs as $slug) {
            $slug = sanitize_html_class(is_scalar($slug) ? (string) $slug : '');

            if ($slug !== '') {
                $clean[$slug] = true;
            }
        }

        $clean = array_keys($clean);
        sort($clean);

        return $clean;
    }
}
