<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Content\ImageSizes;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;
use WP_Post;

/**
 * `[turgee_courses]` - a card grid of the site's published courses, for
 * any page.
 *
 * Each card: thumbnail, title, excerpt, lesson count, whether the course is
 * open or free, and for a signed-in student their progress, with the button
 * reading "Continue" once they have started. Every card links to the
 * course's own page, which decides what a visitor may open.
 *
 * Turgor Exam Engine Pro replaces this grid with its storefront (products,
 * prices, bundles) through the 'turgee_lms_course_catalog_html' filter.
 *
 * Attributes:
 *   limit    how many courses (default 12, at most 100)
 *   orderby  title | date | menu_order (default menu_order, then title)
 *   order    ASC | DESC (default ASC)
 */
final class CourseList
{
    public const HANDLE = 'turgee-course-catalog';

    private const MAX_LIMIT = 100;

    /**
     * @param array<string, mixed>|string $atts
     */
    public static function html($atts, int $userId): string
    {
        $atts = shortcode_atts(
            ['limit' => 12, 'orderby' => 'menu_order', 'order' => 'ASC'],
            is_array($atts) ? $atts : [],
            'turgee_courses'
        );

        $limit   = max(1, min(self::MAX_LIMIT, absint($atts['limit'])));
        $orderby = in_array($atts['orderby'], ['title', 'date', 'menu_order'], true) ? $atts['orderby'] : 'menu_order';
        $order   = strtoupper((string) $atts['order']) === 'DESC' ? 'DESC' : 'ASC';

        $courses = get_posts([
            'post_type'        => Types::course(),
            'post_status'      => 'publish',
            'posts_per_page'   => $limit,
            'orderby'          => $orderby === 'menu_order' ? ['menu_order' => $order, 'title' => 'ASC'] : [$orderby => $order],
            'suppress_filters' => false,
        ]);

        wp_enqueue_style(self::HANDLE, Assets::url() . 'course-catalog.css', [], Assets::version('course-catalog.css'));

        if ($courses === []) {
            return '<p class="tg-catalog__empty">' . esc_html__('No courses yet.', 'turgor-exam-engine') . '</p>';
        }

        $ids      = array_map(static fn (WP_Post $p): int => (int) $p->ID, $courses);
        $lessons  = self::lessonCounts($ids);
        $access   = self::accessModes($ids);
        $progress = $userId > 0 ? self::progress($userId, $ids) : [];

        $html = '<ul class="tg-catalog">';

        foreach ($courses as $course) {
            $html .= self::card($course, $lessons[$course->ID] ?? 0, $access[$course->ID] ?? null, $progress[$course->ID] ?? null);
        }

        return $html . '</ul>';
    }

    /**
     * @param array{access_mode:string, price_type:string}|null $access
     */
    private static function card(WP_Post $course, int $lessonCount, ?array $access, ?int $percent): string
    {
        $url   = (string) get_permalink($course);
        $thumb = get_the_post_thumbnail($course, ImageSizes::COURSE_THUMBNAIL, ['class' => 'tg-catalog__thumb', 'loading' => 'lazy']);

        $meta = [];

        if ($lessonCount > 0) {
            /* translators: %d: number of lessons */
            $meta[] = sprintf(_n('%d lesson', '%d lessons', $lessonCount, 'turgor-exam-engine'), $lessonCount);
        }

        if ($access !== null && $access['access_mode'] === 'open') {
            $meta[] = __('Open to everyone', 'turgor-exam-engine');
        } elseif ($access !== null && $access['price_type'] === 'free') {
            $meta[] = __('Free', 'turgor-exam-engine');
        }

        if ($percent !== null) {
            /* translators: %d: percent of the course completed */
            $meta[] = sprintf(__('%d%% complete', 'turgor-exam-engine'), $percent);
        }

        $cta = $percent !== null && $percent > 0
            ? __('Continue', 'turgor-exam-engine')
            : __('View course', 'turgor-exam-engine');

        return '<li class="tg-catalog__card"' . CardTerms::attribute($course) . '>'
            . '<a class="tg-catalog__link" href="' . esc_url($url) . '">'
            . ($thumb !== '' ? $thumb : '')
            . '<h3 class="tg-catalog__title">' . esc_html(get_the_title($course)) . '</h3>'
            . (has_excerpt($course) ? '<p class="tg-catalog__excerpt">' . esc_html(get_the_excerpt($course)) . '</p>' : '')
            . ($meta !== [] ? '<p class="tg-catalog__price">' . esc_html(implode(' · ', $meta)) . '</p>' : '')
            . '</a>'
            . '<a class="tg-catalog__cta" href="' . esc_url($url) . '">' . esc_html($cta) . '</a>'
            . '</li>';
    }

    /**
     * @param int[] $courseIds
     * @return array<int, int>
     */
    private static function lessonCounts(array $courseIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per course ID passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT course_id, COUNT(*) AS n FROM %i
              WHERE item_type = 'lesson' AND course_id IN ({$placeholders})
              GROUP BY course_id",
            Tables::courseStructure(),
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->course_id] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * @param int[] $courseIds
     * @return array<int, array{access_mode:string, price_type:string}>
     */
    private static function accessModes(array $courseIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per course ID passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT course_id, access_mode, price_type FROM %i WHERE course_id IN ({$placeholders})",
            Tables::courseAccess(),
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $modes = [];

        foreach ($rows as $row) {
            $modes[(int) $row->course_id] = [
                'access_mode' => (string) $row->access_mode,
                'price_type'  => (string) $row->price_type,
            ];
        }

        return $modes;
    }

    /**
     * Percent complete per course, for courses this student has a progress
     * row on.
     *
     * @param int[] $courseIds
     * @return array<int, int>
     */
    private static function progress(int $userId, array $courseIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per course ID passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT course_id, percent FROM %i WHERE user_id = %d AND course_id IN ({$placeholders})",
            Tables::progressCache(),
            $userId,
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $percent = [];

        foreach ($rows as $row) {
            $percent[(int) $row->course_id] = max(0, min(100, (int) $row->percent));
        }

        return $percent;
    }
}
