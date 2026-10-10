<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * How are this site's lessons actually authored?
 *
 * WHY THIS COMES BEFORE ANY CODE
 *
 * `lb_get_lesson_detail()` is the last thing that blocks a route, and it is not
 * LearnDash - it is the live site's own function in lb-app-api.php, running an
 * Elementor pipeline that strips document wrappers and scopes chapter CSS.
 * Replacing it means replacing a renderer, and a renderer is a very different
 * size of job depending on how much of the content actually needs it.
 *
 * If every lesson is an Elementor document, the pipeline is the job. If most
 * are ordinary post_content with an H5P shortcode, then most lessons need
 * `the_content` and nothing more, and the Elementor path is a minority case
 * that can keep deferring to the legacy while the rest moves across.
 *
 * Nobody knows which. That is the whole reason this exists, and the pattern is
 * the one that has paid off repeatedly here: the question bank was assumed
 * post-backed and was 94% not; attempt timestamps were assumed to be starts and
 * were completions. Measuring first has been cheaper than guessing every single
 * time.
 *
 * THE APP-SIDE CONTRACT THIS HAS TO PRESERVE
 *
 * LessonViewModel scans the returned HTML for `action=h5p_embed...id=N` and
 * pulls those slide decks down for a native carousel, then strips the iframes
 * out of the WebView. So the replacement cannot just return post_content: an
 * unrendered `[h5p id="19"]` shortcode produces no iframe, the regex matches
 * nothing, and the carousel silently shows nothing on a lesson that looks fine
 * otherwise. Counting the shortcodes is counting the lessons that would break
 * that way.
 *
 * READ-ONLY.
 */
final class LessonContentSurvey
{
    /** The step types the lesson_detail route serves. */
    private const TYPES = ['sfwd-lessons', 'sfwd-topic'];

    /**
     * @return array{
     *   total:int, by_type:array<string, int>,
     *   elementor:int, elementor_builder:int,
     *   h5p_shortcode:int, h5p_iframe:int,
     *   plain:int, empty:int, both:int,
     *   shortcodes:array<int, array{tag:string, lessons:int}>,
     *   elementor_active:bool, h5p_active:bool
     * }
     */
    public static function run(): array
    {
        global $wpdb;

        $typeHolders = implode(',', array_fill(0, count(self::TYPES), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $typeHolders is only %s markers, one per entry in self::TYPES, each passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_type, p.post_content,
                    (SELECT meta_value FROM %i
                      WHERE post_id = p.ID AND meta_key = '_elementor_data' LIMIT 1) AS elementor,
                    (SELECT meta_value FROM %i
                      WHERE post_id = p.ID AND meta_key = '_elementor_edit_mode' LIMIT 1) AS edit_mode
               FROM %i p
              WHERE p.post_type IN ({$typeHolders})
                AND p.post_status = 'publish'",
            $wpdb->postmeta,
            $wpdb->postmeta,
            $wpdb->posts,
            ...self::TYPES
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $result = [
            'total'             => count($rows),
            'by_type'           => [],
            'elementor'         => 0,
            'elementor_builder' => 0,
            'h5p_shortcode'     => 0,
            'h5p_iframe'        => 0,
            'plain'             => 0,
            'empty'             => 0,
            'both'              => 0,
            'nothing_at_all'    => 0,
            'nothing_at_all_ids' => [],
            'builder_without_data' => 0,
            'builder_without_data_ids' => [],
            'shortcodes'        => [],
            'elementor_active'  => defined('ELEMENTOR_VERSION') || class_exists('\Elementor\Plugin'),
            'h5p_active'        => defined('H5P_VERSION') || class_exists('H5P_Plugin'),
        ];

        $shortcodeCounts = [];

        foreach ($rows as $row) {
            $type    = (string) $row->post_type;
            $content = (string) $row->post_content;
            $trimmed = trim($content);

            $result['by_type'][$type] = ($result['by_type'][$type] ?? 0) + 1;

            // An Elementor document is one with a non-empty _elementor_data
            // blob. The edit mode is counted separately because a page can
            // carry leftover data from a builder that is no longer driving it,
            // and treating those as Elementor documents would overstate the
            // work.
            $hasElementor = is_string($row->elementor) && trim($row->elementor) !== ''
                && trim($row->elementor) !== '[]';

            if ($hasElementor) {
                $result['elementor']++;
            }

            if ((string) $row->edit_mode === 'builder') {
                $result['elementor_builder']++;
            }

            if ($trimmed === '') {
                $result['empty']++;

                // NOTHING TO RENDER, from either source.
                //
                // The live survey put 69 of 219 lessons here - almost a third -
                // and it took subtracting three published totals to see it.
                // Either they are placeholders, or their body lives somewhere
                // neither column looks, and the second would mean a replacement
                // that reads both columns still serves a blank page. Counted
                // outright rather than left to arithmetic.
                if (! $hasElementor) {
                    $result['nothing_at_all']++;
                    $result['nothing_at_all_ids'][] = (int) $row->ID;
                }
            } elseif (! $hasElementor) {
                $result['plain']++;
            } else {
                $result['both']++;
            }

            // Marked as Elementor-built with no Elementor data behind it.
            //
            // The live survey reported 84 in builder mode against 82 with data,
            // and a count that exceeds its own superset is worth naming: those
            // two lessons would render blank through an Elementor pipeline and
            // fine through the_content, so which path they take decides whether
            // they work.
            if ((string) $row->edit_mode === 'builder' && ! $hasElementor) {
                $result['builder_without_data']++;
                $result['builder_without_data_ids'][] = (int) $row->ID;
            }

            // Two different H5P shapes, and they need different handling. A
            // SHORTCODE has to be run through do_shortcode or the app's regex
            // finds nothing; an IFRAME is already rendered and survives being
            // passed through untouched.
            if (preg_match('/\[h5p\b/i', $content) === 1) {
                $result['h5p_shortcode']++;
            }

            if (stripos($content, 'action=h5p_embed') !== false) {
                $result['h5p_iframe']++;
            }

            foreach (self::shortcodeTags($content) as $tag) {
                $shortcodeCounts[$tag] = ($shortcodeCounts[$tag] ?? 0) + 1;
            }
        }

        arsort($shortcodeCounts);

        foreach (array_slice($shortcodeCounts, 0, 20, true) as $tag => $count) {
            $result['shortcodes'][] = ['tag' => (string) $tag, 'lessons' => (int) $count];
        }

        return $result;
    }

    /**
     * Every distinct shortcode tag in one lesson.
     *
     * Not just H5P. Anything unrendered in the body is something the
     * replacement has to put through the shortcode pipeline, and a tag nobody
     * remembered - an exam embed, a slider, a video player - is exactly the
     * kind of thing that turns "return the content" into a support ticket.
     *
     * @return string[]
     */
    private static function shortcodeTags(string $content): array
    {
        if (preg_match_all('/\[([a-z][a-z0-9_-]*)[\s\]\/]/i', $content, $matches) === false) {
            return [];
        }

        // Markdown-style link text and stray brackets produce false positives,
        // so anything WordPress does not recognise as a registered shortcode is
        // dropped - except h5p and lem_exam, which are registered by plugins
        // that may not be loaded in the context this runs from.
        $known = ['h5p', 'lem_exam'];

        return array_values(array_unique(array_filter(
            array_map('strtolower', $matches[1]),
            static fn (string $tag): bool => in_array($tag, $known, true) || shortcode_exists($tag)
        )));
    }
}
