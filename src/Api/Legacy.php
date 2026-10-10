<?php
declare(strict_types=1);

namespace Turgor\LMS\Api;

if (! defined('ABSPATH')) {
    exit;
}

use WP_Error;
use WP_REST_Request;

/**
 * The one place that knows lb-app-api.php's function names.
 *
 * WHY CALL THE LEGACY CODE AT ALL
 *
 * Some of what the app needs is not in the tg_* tables and should not be. The
 * lesson body is the clearest case: `lb_get_lesson_detail()` does not read
 * `post_content` - it explicitly avoids it, with a comment recording that
 * post_content was confirmed stale and missing the `.tg-card` wrappers, because
 * Elementor's real source is `_elementor_data`. It then runs the result through
 * H5P shortcode rewriting in two forms, full-document wrapper stripping,
 * per-chapter CSS scoping with `var()` resolution, SVG protection around
 * wpautop(), a heading-renumbering pass, and ~150 lines of injected stylesheet -
 * carrying at least four separately-debugged fixes, each with its reasoning in
 * the file.
 *
 * Reimplementing that to serve a route is not migration work, it is rewriting a
 * rendering pipeline nobody asked to change, and the failure mode is a lesson
 * whose diagrams silently stop rendering on a student's phone.
 *
 * IN-PROCESS, NOT INTERCEPTED
 *
 * This calls the PHP function directly. The rejected alternative was
 * `rest_post_dispatch`, which runs the whole legacy handler and then discards
 * or replaces its response - so the new code could only ever ADD time. Here the
 * legacy work happens exactly once, only for the parts we cannot yet produce,
 * and everything else comes from tg_*.
 *
 * ONE PLACE, SO IT CAN BE DELETED FROM ONE PLACE
 *
 * Every dependency on the unversioned live file is a name in this class. When
 * sub-project #7 models products, `courses()` goes; when the content pipeline
 * moves into the plugin, `lessonDetail()` goes. Scattering `function_exists()`
 * through the handlers would make that a search-and-hope.
 */
final class Legacy
{
    public const LESSON_DETAIL = 'lb_get_lesson_detail';
    public const DASHBOARD_DATA = 'LB_Dashboard_Data';

    /**
     * Whether the legacy function backing a route is loaded.
     *
     * Checked rather than assumed. lb-app-api.php is not in any repository and
     * is edited over cPanel, so "it is always there" is a statement about
     * today.
     */
    public static function has(string $function): bool
    {
        return function_exists($function);
    }

    /**
     * The dashboard payload, in full.
     *
     * `LB_Dashboard_Data::get_user_summary()` and NOT `get_website_summary()`.
     * The two exist precisely so website-only additions cannot reach the app,
     * and its own docblock calls the first one the frozen, app-facing contract.
     * Calling the wrong one would send the app fields its DTOs have never seen -
     * harmless today, and exactly the kind of thing that stops being harmless
     * quietly.
     *
     * Everything except `my_courses` is passed through untouched. The analytics
     * - total_tests, average_score, score_distribution, series[], topics[],
     * leaderboard[], percentile - are computed from the WpProQuiz schema and
     * belong to sub-project #4. Synthesising them here would mean either
     * blocking this route on the quiz engine or shipping empty analytics to a
     * live app.
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function dashboardSummary(int $userId)
    {
        if (! class_exists(self::DASHBOARD_DATA)) {
            return new WP_Error(
                'tg_legacy_unavailable',
                'The dashboard data class is not loaded. Hand the dashboard_summary route '
                . 'back until it is present again.',
                ['status' => 503]
            );
        }

        /** @var array<string, mixed> $summary */
        $summary = call_user_func([self::DASHBOARD_DATA, 'get_user_summary'], $userId);

        return is_array($summary)
            ? $summary
            : new WP_Error(
                'tg_legacy_unreadable',
                'The dashboard data class returned something unexpected.',
                ['status' => 502]
            );
    }

    /**
     * The rendered lesson: content, has_h5p, view_url.
     *
     * Returns the legacy array untouched, or a WP_Error the caller should
     * return as-is. It deliberately does NOT substitute a fallback body: a
     * lesson rendered from `post_content` would be missing its wrappers and its
     * styles, and would look like a broken lesson rather than a broken server.
     * A 503 is honest and reversible; a silently degraded lesson is neither.
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function lessonDetail(WP_REST_Request $request)
    {
        if (! self::has(self::LESSON_DETAIL)) {
            return new WP_Error(
                'tg_legacy_unavailable',
                'The lesson content pipeline is not loaded. Unclaim the lesson_detail route '
                . 'until lb-app-api.php is present again.',
                ['status' => 503]
            );
        }

        /** @var array<string, mixed>|WP_Error $result */
        $result = call_user_func(self::LESSON_DETAIL, $request);

        return $result;
    }
}
