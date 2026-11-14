<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuizPool;
use Turgor\LMS\Write\QuizSettings;
use WP_Post;

/**
 * `[turgee_quizzes]` - a card grid of the site's standalone mock tests, for
 * any page.
 *
 * Lists the published quizzes ticked "Open to every signed-in student" in
 * their settings: the ones any student can sit from their own page. A quiz
 * that only opens inside its course is not listed - a student could not
 * take it from here.
 *
 * Each card: title, excerpt, question count, time limit, whether wrong
 * answers lose marks, and for a signed-in student their best score, with
 * the button reading Start, Resume or Retake.
 *
 * Attributes:
 *   limit    how many quizzes (default 12, at most 100)
 *   orderby  date | title | menu_order (default date)
 *   order    ASC | DESC (default DESC - newest first)
 *
 * Same markup and stylesheet as CourseList, so the two grids match.
 */
final class QuizList
{
    private const MAX_LIMIT = 100;

    /**
     * @param array<string, mixed>|string $atts
     */
    public static function html($atts, int $userId): string
    {
        $atts = shortcode_atts(
            ['limit' => 12, 'orderby' => 'date', 'order' => 'DESC'],
            is_array($atts) ? $atts : [],
            'turgee_quizzes'
        );

        $limit   = max(1, min(self::MAX_LIMIT, absint($atts['limit'])));
        $orderby = in_array($atts['orderby'], ['title', 'date', 'menu_order'], true) ? $atts['orderby'] : 'date';
        $order   = strtoupper((string) $atts['order']) === 'ASC' ? 'ASC' : 'DESC';

        wp_enqueue_style(CourseList::HANDLE, Assets::url() . 'course-catalog.css', [], Assets::version('course-catalog.css'));

        $open = self::openQuizzes();

        $quizzes = $open === [] ? [] : get_posts([
            'post_type'        => Types::quiz(),
            'post_status'      => 'publish',
            'post__in'         => array_keys($open),
            'posts_per_page'   => $limit,
            'orderby'          => [$orderby => $order, 'ID' => $order],
            'suppress_filters' => false,
        ]);

        if ($quizzes === []) {
            return '<p class="tg-catalog__empty">' . esc_html__('No mock tests yet.', 'turgor-exam-engine') . '</p>';
        }

        $ids      = array_map(static fn (WP_Post $p): int => (int) $open[(int) $p->ID]['id'], $quizzes);
        $counts   = self::questionCounts($ids);
        $attempts = $userId > 0 ? self::attempts($userId, $ids) : [];

        $html = '<ul class="tg-catalog tg-catalog--quizzes">';

        foreach ($quizzes as $quiz) {
            $row = $open[(int) $quiz->ID];

            $html .= self::card($quiz, $row, $counts[$row['id']] ?? 0, $attempts[$row['id']] ?? null);
        }

        return $html . '</ul>';
    }

    /**
     * @param array{id:int, time_limit:?int, negative:bool}                  $row
     * @param array{best:?float, max:?float, done:int, open:int}|null        $attempts
     */
    private static function card(WP_Post $quiz, array $row, int $questions, ?array $attempts): string
    {
        $url  = (string) get_permalink($quiz);
        $meta = [];

        /* translators: %d: number of questions */
        $meta[] = sprintf(_n('%d question', '%d questions', $questions, 'turgor-exam-engine'), $questions);

        if ($row['time_limit'] !== null && $row['time_limit'] > 0) {
            $minutes = (int) ceil($row['time_limit'] / 60);

            /* translators: %d: time limit in minutes */
            $meta[] = sprintf(_n('%d minute', '%d minutes', $minutes, 'turgor-exam-engine'), $minutes);
        }

        if ($row['negative']) {
            $meta[] = __('Negative marking', 'turgor-exam-engine');
        }

        $result = '';

        if ($attempts !== null && $attempts['done'] > 0 && $attempts['best'] !== null) {
            $result = sprintf(
                /* translators: 1: best score, 2: maximum score */
                __('Your best: %1$s / %2$s', 'turgor-exam-engine'),
                self::number($attempts['best']),
                self::number((float) $attempts['max'])
            );
        }

        if ($attempts !== null && $attempts['open'] > 0) {
            $cta = __('Resume', 'turgor-exam-engine');
        } elseif ($attempts !== null && $attempts['done'] > 0) {
            $cta = __('Retake', 'turgor-exam-engine');
        } else {
            $cta = __('Start test', 'turgor-exam-engine');
        }

        return '<li class="tg-catalog__card"' . CardTerms::attribute($quiz) . '>'
            . '<a class="tg-catalog__link" href="' . esc_url($url) . '">'
            . '<h3 class="tg-catalog__title">' . esc_html(get_the_title($quiz)) . '</h3>'
            . (has_excerpt($quiz) ? '<p class="tg-catalog__excerpt">' . esc_html(get_the_excerpt($quiz)) . '</p>' : '')
            // One chip each - "10 minutes" and "Negative marking" are facts a
            // student compares between tests, and a single dotted sentence
            // made them read as one.
            . '<p class="tg-catalog__price tg-catalog__chips">'
            . implode('', array_map(
                static fn (string $fact): string => '<span class="tg-catalog__chip">' . esc_html($fact) . '</span>',
                $meta
            ))
            . '</p>'
            . ($result !== '' ? '<p class="tg-catalog__price tg-catalog__result">' . esc_html($result) . '</p>' : '')
            . '</a>'
            . '<a class="tg-catalog__cta" href="' . esc_url($url) . '">' . esc_html($cta) . '</a>'
            . '</li>';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format_i18n($value, 2), '0'), '.,');
    }

    /**
     * Quizzes open to every signed-in student, keyed by quiz post ID, with
     * what each card needs from turgee_quizzes.
     *
     * @return array<int, array{id:int, time_limit:?int, negative:bool}>
     */
    private static function openQuizzes(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, quiz_post_id, time_limit, uses_default_time_limit, negative_marking
               FROM %i
              WHERE open_to_all = 1 AND quiz_post_id IS NOT NULL',
            Tables::quizzes()
        ));

        $default = QuizSettings::defaults()['time_limit'] ?? null;
        $open    = [];

        foreach ($rows as $row) {
            $limit = (int) $row->uses_default_time_limit === 1 ? $default : $row->time_limit;

            $open[(int) $row->quiz_post_id] = [
                'id'         => (int) $row->id,
                'time_limit' => $limit === null || $limit === '' ? null : (int) $limit,
                'negative'   => (int) $row->negative_marking === 1,
            ];
        }

        return $open;
    }

    /**
     * @param int[] $quizIds turgee_quizzes.id
     * @return array<int, int>
     */
    private static function questionCounts(array $quizIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($quizIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per quiz ID passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT quiz_id, COUNT(*) AS n FROM %i WHERE quiz_id IN ({$placeholders}) GROUP BY quiz_id",
            Tables::quizQuestions(),
            ...$quizIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->quiz_id] = (int) $row->n;
        }

        // A quiz with a question pool asks what its pools can give as well as
        // what is placed on it; the plain count above would understate it.
        foreach ($quizIds as $quizId) {
            if (QuizPool::has((int) $quizId)) {
                $counts[(int) $quizId] = QuizPool::questionCount((int) $quizId);
            }
        }

        return $counts;
    }

    /**
     * This student's attempts per quiz: best submitted score, and whether
     * one is still open.
     *
     * @param int[] $quizIds turgee_quizzes.id
     * @return array<int, array{best:?float, max:?float, done:int, open:int}>
     */
    private static function attempts(int $userId, array $quizIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($quizIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per quiz ID passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT quiz_id,
                    MAX(CASE WHEN status <> 'in_progress' THEN score END)     AS best,
                    MAX(CASE WHEN status <> 'in_progress' THEN max_score END) AS max,
                    SUM(status <> 'in_progress')                             AS done,
                    SUM(status = 'in_progress')                              AS open
               FROM %i
              WHERE user_id = %d AND quiz_id IN ({$placeholders})
              GROUP BY quiz_id",
            Tables::attempts(),
            $userId,
            ...$quizIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $attempts = [];

        foreach ($rows as $row) {
            $attempts[(int) $row->quiz_id] = [
                'best' => $row->best === null ? null : (float) $row->best,
                'max'  => $row->max === null ? null : (float) $row->max,
                'done' => (int) $row->done,
                'open' => (int) $row->open,
            ];
        }

        return $attempts;
    }
}
